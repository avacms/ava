<?php

declare(strict_types=1);

namespace Ava\Tests\Routing;

use Ava\Http\Request;
use Ava\Http\Response;
use Ava\Routing\RouteMatch;
use Ava\Routing\Router;
use Ava\Testing\TestCase;

/**
 * Tests for the Router class.
 * 
 * These tests use dependency injection to test routing behavior
 * with the real application instance.
 */
final class RouterTest extends TestCase
{
    private Router $router;
    private bool $originalTrailingSlash;

    public function setUp(): void
    {
        // Extension-route tests must not inherit a site's canonical URL policy:
        // trailing-slash redirects intentionally run before exact system routes.
        $ref = new \ReflectionProperty($this->app, 'config');
        $ref->setAccessible(true);
        $config = $ref->getValue($this->app);
        $this->originalTrailingSlash = (bool) ($config['routing']['trailing_slash'] ?? false);
        $config['routing']['trailing_slash'] = false;
        $ref->setValue($this->app, $config);

        $this->router = $this->app->router();
    }

    public function tearDown(): void
    {
        $ref = new \ReflectionProperty($this->app, 'config');
        $ref->setAccessible(true);
        $config = $ref->getValue($this->app);
        $config['routing']['trailing_slash'] = $this->originalTrailingSlash;
        $ref->setValue($this->app, $config);
    }

    /**
     * Create a request for testing.
     */
    private function createRequest(string $path, string $method = 'GET', array $query = []): Request
    {
        return new Request($method, $path, $query);
    }

    public function testExactRoutePreservesContentKeyWhenReparsingItem(): void
    {
        $method = new \ReflectionMethod($this->router, 'handleExactRoute');
        $method->setAccessible(true);

        $match = $method->invoke(
            $this->router,
            [
                'type' => 'single',
                'content_type' => 'page',
                'content_key' => '',
                'file' => 'pages/index.md',
                'template' => 'page.php',
            ],
            $this->app->repository(),
            $this->createRequest('/')
        );

        $this->assertNotNull($match);
        $this->assertSame('', $match->getContentItem()?->contentKey());
    }

    // =========================================================================
    // System Routes (addRoute)
    // =========================================================================

    public function testAddRouteRegistersExactRoute(): void
    {
        $called = false;
        $this->router->addRoute('/test-exact', function ($request) use (&$called) {
            $called = true;
            return new Response('OK');
        });

        $request = $this->createRequest('/test-exact');
        $match = $this->router->match($request);

        $this->assertTrue($called);
        $this->assertNotNull($match);
        $this->assertEquals('plugin', $match->getType());
    }

    public function testAddRouteWithParameterPlaceholders(): void
    {
        $capturedParams = [];
        $this->router->addRoute('/api/items/{id}', function ($request, $params) use (&$capturedParams) {
            $capturedParams = $params;
            return new Response('OK');
        });

        $request = $this->createRequest('/api/items/123');
        $match = $this->router->match($request);

        $this->assertNotNull($match);
        $this->assertEquals('123', $capturedParams['id']);
    }

    public function testAddRouteWithMultiplePlaceholders(): void
    {
        $capturedParams = [];
        $this->router->addRoute('/api/{type}/{id}', function ($request, $params) use (&$capturedParams) {
            $capturedParams = $params;
            return new Response('OK');
        });

        $request = $this->createRequest('/api/posts/456');
        $match = $this->router->match($request);

        $this->assertNotNull($match);
        $this->assertEquals('posts', $capturedParams['type']);
        $this->assertEquals('456', $capturedParams['id']);
    }

    public function testAddRouteDoesNotMatchPartialPath(): void
    {
        $called = false;
        $this->router->addRoute('/test', function () use (&$called) {
            $called = true;
            return new Response('OK');
        });

        $request = $this->createRequest('/test/extra');
        $this->router->match($request);

        $this->assertFalse($called);
    }

    // =========================================================================
    // Prefix Routes (addPrefixRoute)
    // =========================================================================

    public function testAddPrefixRouteMatchesPrefix(): void
    {
        $called = false;
        // Use a unique path that won't conflict with other routes
        $this->router->addPrefixRoute('/api-test-prefix-v1/', function ($request) use (&$called) {
            $called = true;
            return new Response('OK');
        });

        $request = $this->createRequest('/api-test-prefix-v1/users');
        $match = $this->router->match($request);

        $this->assertTrue($called);
        $this->assertNotNull($match);
    }

    public function testAddPrefixRouteMatchesMultiplePaths(): void
    {
        $paths = [];
        // Use a unique prefix path
        $this->router->addPrefixRoute('/unique-prefix-test/', function ($request) use (&$paths) {
            $paths[] = $request->path();
            return new Response('OK');
        });

        $this->router->match($this->createRequest('/unique-prefix-test/one'));
        $this->router->match($this->createRequest('/unique-prefix-test/two/three'));

        $this->assertCount(2, $paths);
        $this->assertContains('/unique-prefix-test/one', $paths);
        $this->assertContains('/unique-prefix-test/two/three', $paths);
    }

    // =========================================================================
    // Route Handler Return Types
    // =========================================================================

    public function testHandlerReturningResponseCreatesPluginMatch(): void
    {
        $this->router->addRoute('/response-test', function () {
            return new Response('Direct response', 200);
        });

        $request = $this->createRequest('/response-test');
        $match = $this->router->match($request);

        $this->assertNotNull($match);
        $this->assertEquals('plugin', $match->getType());
        $this->assertEquals('__raw__', $match->getTemplate());
    }

    public function testHandlerReturningRouteMatchPassesThrough(): void
    {
        $this->router->addRoute('/match-test', function () {
            return new RouteMatch(
                type: 'custom',
                template: 'custom.php',
                params: ['custom' => true]
            );
        });

        $request = $this->createRequest('/match-test');
        $match = $this->router->match($request);

        $this->assertNotNull($match);
        $this->assertEquals('custom', $match->getType());
        $this->assertEquals('custom.php', $match->getTemplate());
    }

    public function testHandlerReturningNullReturnsNull(): void
    {
        $this->router->addRoute('/null-test', function () {
            return null;
        });

        $request = $this->createRequest('/null-test');
        $match = $this->router->match($request);

        // Handler returned null, but system routes matched, so we get null back
        $this->assertNull($match);
    }

    // =========================================================================
    // URL Generation
    // =========================================================================

    public function testUrlForReturnsUrlForExistingContent(): void
    {
        // The hello-world post should exist in the test content
        $url = $this->router->urlFor('post', 'hello-world');

        // If content exists, we should get a URL back
        if ($url !== null) {
            $this->assertStringContains('/hello-world', $url);
        } else {
            // If content index isn't built, URL will be null - skip assertion
            $this->markSkipped('Content index not available');
        }
    }

    public function testUrlForReturnsNullForNonexistentContent(): void
    {
        $url = $this->router->urlFor('post', 'nonexistent-slug-12345');
        $this->assertNull($url);
    }

    // =========================================================================
    // Route Priority
    // =========================================================================

    public function testPrefixRoutesMatchBeforeSystemRoutes(): void
    {
        // Prefix routes run before system routes so that namespaced handlers
        // (e.g. /theme/, /api/) can never be blocked by an overlapping exact route.
        $matchedRoute = null;

        $this->router->addPrefixRoute('/priority/', function () use (&$matchedRoute) {
            $matchedRoute = 'prefix';
            return new Response('prefix');
        });

        $this->router->addRoute('/priority/exact', function () use (&$matchedRoute) {
            $matchedRoute = 'exact';
            return new Response('exact');
        });

        $request = $this->createRequest('/priority/exact');
        $this->router->match($request);

        $this->assertEquals('prefix', $matchedRoute);
    }

    public function testPrefixRoutesAreExemptFromTrailingSlashRedirect(): void
    {
        // When trailing_slash enforcement is enabled, prefix routes must still
        // be served without a redirect — they own their URL namespace and must
        // not have content-level URL canonicalization applied to them.
        // (Regression: assets under /theme/ were being 301-redirected to
        //  /theme/style.css/ when routing.trailing_slash = true.)
        $ref = new \ReflectionProperty($this->app, 'config');
        $ref->setAccessible(true);
        $config = $ref->getValue($this->app);
        $original = $config['routing']['trailing_slash'] ?? false;
        $config['routing']['trailing_slash'] = true;
        $ref->setValue($this->app, $config);

        try {
            $served = false;
            $this->router->addPrefixRoute('/static-assets/', function () use (&$served) {
                $served = true;
                return new Response('asset content');
            });

            // Path has no trailing slash — without the fix this would redirect.
            $request = $this->createRequest('/static-assets/app.css');
            $match = $this->router->match($request);

            $this->assertTrue($served, 'Prefix route handler was not called — likely intercepted by trailing slash redirect');
            $this->assertNotNull($match);
            $this->assertNotEquals('redirect', $match->getType());
        } finally {
            $config['routing']['trailing_slash'] = $original;
            $ref->setValue($this->app, $config);
        }
    }

    // =========================================================================
    // Archive Sorting
    // =========================================================================

    public function testArchiveRouteAppliesContentTypeSorting(): void
    {
        // The /blog archive should exist for the 'post' content type (sorting: date_desc)
        $request = $this->createRequest('/blog');
        $match = $this->router->match($request);

        if ($match === null || $match->getType() !== 'archive') {
            $this->markSkipped('Blog archive route not available');
            return;
        }

        $query = $match->getQuery();
        $this->assertNotNull($query);

        // post type has sorting: date_desc
        $this->assertEquals('date', $query->getOrderBy());
        $this->assertEquals('desc', $query->getOrder());
    }

    public function testArchiveQueryParamsDoNotOverrideSortingByDefault(): void
    {
        // Archive with pagination params, but no orderby override
        $request = $this->createRequest('/blog', 'GET', ['paged' => '1']);
        $match = $this->router->match($request);

        if ($match === null || $match->getType() !== 'archive') {
            $this->markSkipped('Blog archive route not available');
            return;
        }

        $query = $match->getQuery();
        $this->assertNotNull($query);

        // Should still have content type sorting
        $this->assertEquals('date', $query->getOrderBy());
        $this->assertEquals('desc', $query->getOrder());
    }

    public function testArchivePagesPastTheLastPageAreNotFound(): void
    {
        // ?paged accepts values up to Query::MAX_PAGE, and every one past the
        // end used to render an empty archive: an unbounded supply of requests
        // that scan the index and can never be cached. They 404 instead.
        $archive = $this->router->match($this->createRequest('/blog'));
        if ($archive === null || $archive->getType() !== 'archive') {
            $this->markSkipped('Blog archive route not available');
            return;
        }

        $firstEmptyPage = max(1, $archive->getQuery()->totalPages()) + 1;

        $this->assertNull($this->router->match(
            $this->createRequest('/blog', 'GET', ['paged' => (string) $firstEmptyPage])
        ));
        $this->assertNull($this->router->match(
            $this->createRequest('/blog', 'GET', ['paged' => '999999'])
        ));

        // An empty archive is still a real page one.
        $this->assertNotNull($this->router->match(
            $this->createRequest('/blog', 'GET', ['paged' => '1'])
        ));
    }

    public function testContentRoutesRejectMethodsOtherThanGetAndHead(): void
    {
        foreach (['POST', 'DELETE', 'OPTIONS'] as $method) {
            $match = $this->router->match($this->createRequest('/', $method));

            $this->assertNotNull($match);
            $this->assertTrue($match->hasResponse());
            $this->assertEquals(405, $match->getResponse()->status());
            $this->assertEquals('GET, HEAD', $match->getResponse()->header('Allow'));
        }

        $head = $this->router->match($this->createRequest('/', 'HEAD'));
        $this->assertNotNull($head);
        $this->assertFalse($head->hasResponse());
    }

    public function testPluginRoutesStillReceiveOtherMethods(): void
    {
        $this->router->addRoute('/method-test', fn(Request $request) => new Response($request->method(), 200));

        $match = $this->router->match($this->createRequest('/method-test', 'POST'));

        $this->assertNotNull($match);
        $this->assertEquals('plugin', $match->getType());
    }

    public function testContentMethodsAreConfigurable(): void
    {
        $ref = new \ReflectionProperty($this->app, 'config');
        $ref->setAccessible(true);
        $original = $ref->getValue($this->app);
        $config = $original;
        $config['routing']['content_methods'] = ['GET', 'HEAD', 'post'];
        $ref->setValue($this->app, $config);

        try {
            $match = $this->router->match($this->createRequest('/', 'POST'));
            $this->assertNotNull($match);
            $this->assertFalse($match->hasResponse());
        } finally {
            $ref->setValue($this->app, $original);
        }
    }

    // =========================================================================
    // Open Redirect Protection
    // =========================================================================

    public function testTrailingSlashRedirectDoesNotLeakProtocolRelativeTarget(): void
    {
        // Enforce trailing slashes so a no-slash path triggers a 301 redirect.
        $ref = new \ReflectionProperty($this->app, 'config');
        $ref->setAccessible(true);
        $config = $ref->getValue($this->app);
        $original = $config['routing']['trailing_slash'] ?? false;
        $config['routing']['trailing_slash'] = true;
        $ref->setValue($this->app, $config);

        try {
            // Each of these leading slash/backslash runs would, before the fix,
            // produce a Location header that browsers treat as an off-site,
            // protocol-relative URL (e.g. //evil.com => http://evil.com).
            foreach (['//evil.com', '/\\evil.com', '\\/evil.com', '\\\\evil.com'] as $hostile) {
                $match = $this->router->match($this->createRequest($hostile));

                if ($match === null || $match->getType() !== 'redirect') {
                    continue;
                }

                $target = $match->getRedirectUrl();
                $this->assertNotNull($target);
                // Must be a single-slash, same-origin path.
                $this->assertStringStartsWith('/', $target);
                $this->assertFalse(
                    str_starts_with($target, '//') || str_starts_with($target, '/\\'),
                    'Redirect target is protocol-relative (open redirect): ' . $target
                );
            }
        } finally {
            $config['routing']['trailing_slash'] = $original;
            $ref->setValue($this->app, $config);
        }
    }
}
