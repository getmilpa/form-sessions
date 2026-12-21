<?php

/**
 * This file is part of milpa/form-sessions.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/form-sessions
 */

declare(strict_types=1);

namespace Milpa\FormSessions\Tests;

use Milpa\FormSessions\FormFlow;
use Milpa\WebSecurity\InMemoryCsrfTokenStore;
use PHPUnit\Framework\Attributes\DataProvider;
use Milpa\WebSecurity\PathMatcher;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Use the shipped composition and the actual middleware, including token extraction. */
final class RoutesTest extends StorageCase
{
    private int $constructed = 0;

    private function routes(): RequestHandlerInterface
    {
        $factory = require dirname(__DIR__) . '/config/routes.php';
        $fallback = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };
        return $factory(
            new PathMatcher(['/join'], ['/join/help']),
            $fallback,
            function (): RequestHandlerInterface {
                $this->constructed++;
                $this->store = $this->adapter(true);
                return $this->endpoint();
            },
            new InMemoryCsrfTokenStore(),
            $this->factory,
        );
    }

    /** Keep one endpoint per factory. Neither defining a flow nor touching SQLite is required off route. */
    #[DataProvider('adapters')]
    public function testEndpointFactoryDefersConstructionAndKeepsItsStore(bool $sqlite): void
    {
        $build = require dirname(__DIR__) . '/config/endpoint.php';
        $define = function (): FormFlow {
            $this->constructed++;
            return self::flow();
        };
        $endpoint = $build($define, $this->time, $this->factory, $this->record(...), $sqlite ? $this->path : null);
        self::assertSame(0, $this->constructed);
        self::assertFileDoesNotExist($this->path);
        $handler = $endpoint();
        self::assertSame(1, $this->constructed);
        self::assertFileDoesNotExist($this->path);
        $first = self::controls($this->send('GET', handler: $handler), 'who');
        self::assertSame($handler, $endpoint());
        self::assertSame($sqlite, is_file($this->path));
        $second = $this->send('POST', $first + ['name' => 'Ada'], handler: $endpoint());
        self::assertSame('plan', self::controls($second, 'plan')['_step']);
        self::assertSame(1, $this->constructed);
        $independent = $build($define, $this->time, $this->factory, $this->record(...), null);
        self::assertNotSame($handler, $independent());
        $this->send('GET', ['_draft' => $first['_draft']], handler: $independent(), status: 409);
    }

    /** The explicit prefix excludes lookalikes and permits application exceptions. */
    public function testUnmatchedRoutesSkipAllConstruction(): void
    {
        $routes = $this->routes();
        foreach (['/', '/ping', '/joinery', '/join/help', '/join/help/one'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $response = $routes->handle(new ServerRequest($method, $path));
                self::assertSame(204, $response->getStatusCode());
                self::assertFalse($response->hasHeader('Set-Cookie'));
            }
        }
        self::assertSame(0, $this->constructed);
        self::assertSame([], glob($this->dir . '/*'));
    }

    /** An unsafe request without a session must not even open SQLite. */
    public function testMissingSessionStopsBeforeEndpoint(): void
    {
        $response = $this->routes()->handle(new ServerRequest('POST', '/join'));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(0, $this->constructed);
        self::assertFileDoesNotExist($this->path);
    }

    /** CSRF middleware, session attributes and hardened responses compose across all requests. */
    public function testCsrfRoundTripAndCookiePolicy(): void
    {
        $routes = $this->routes();
        $get = $routes->handle(new ServerRequest('GET', '/join/now'));
        self::assertSame('nosniff', $get->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('DENY', $get->getHeaderLine('X-Frame-Options'));
        $cookie = $get->getHeaderLine('Set-Cookie');
        self::assertSame(1, preg_match('/^__Host-milpa_session=([a-f0-9]{32}); Path=\/; Secure; HttpOnly; SameSite=Lax$/', $cookie, $match));
        $first = self::controls($get, 'who');
        $post = (new ServerRequest('POST', '/join/now'))->withCookieParams(['__Host-milpa_session' => $match[1] ?? throw new \LogicException('Missing session cookie.')]);
        $invalid = $post->withParsedBody(['_csrf' => 'invalid'] + $first + ['name' => 'bad']);
        self::assertSame(403, $routes->handle($invalid)->getStatusCode());
        self::assertSame(1, $this->constructed);
        $second = self::controls($routes->handle($post->withParsedBody($first + ['name' => 'Ada'])), 'plan');
        $third = self::controls($routes->handle($post->withParsedBody($second + ['count' => '2'])), 'when');
        $review = self::controls($routes->handle($post->withParsedBody($third + ['days' => '4'])), '@commit');
        $submit = $post->withParsedBody($review);
        self::assertSame(403, $routes->handle($submit->withHeader('X-CSRF-Token', 'wrong'))->getStatusCode());
        self::assertSame([], $this->records);
        self::assertSame(201, $routes->handle($submit)->getStatusCode());
        self::assertSame(409, $routes->handle($submit)->getStatusCode());
        self::assertCount(1, $this->records);
    }
}
