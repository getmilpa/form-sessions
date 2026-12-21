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

use Milpa\WebSecurity\CsrfMiddleware;
use Milpa\WebSecurity\CsrfTokenStoreInterface;
use Milpa\WebSecurity\OpaqueSessionMiddleware;
use Milpa\WebSecurity\PathMatcher;
use Milpa\WebSecurity\SessionHardeningMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route before constructing the form handler. Share the CSRF store across requests.
 *
 * @param Closure(): RequestHandlerInterface $endpoint
 */
return static function (
    PathMatcher $paths,
    RequestHandlerInterface $fallback,
    Closure $endpoint,
    CsrfTokenStoreInterface $csrf,
    ResponseFactoryInterface $responses,
): RequestHandlerInterface {
    $handler = new class ($endpoint) implements RequestHandlerInterface {
        /** @param Closure(): RequestHandlerInterface $create */
        public function __construct(private readonly Closure $create)
        {
        }

        /** Create the endpoint after CSRF verification. */
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return ($this->create)()->handle($request);
        }
    };
    $middleware = [
        new OpaqueSessionMiddleware(matcher: $paths),
        new SessionHardeningMiddleware(matcher: $paths),
        new CsrfMiddleware($csrf, $responses, matcher: $paths),
    ];
    foreach (array_reverse($middleware) as $layer) {
        $handler = new class ($layer, $handler) implements RequestHandlerInterface {
            /** Wrap the next handler in one PSR-15 middleware. */
            public function __construct(
                private readonly MiddlewareInterface $layer,
                private readonly RequestHandlerInterface $next,
            ) {
            }

            /** Pass the request augmented by the preceding layer. */
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->layer->process($request, $this->next);
            }
        };
    }

    return new class ($paths, $handler, $fallback) implements RequestHandlerInterface {
        /** Bind an opt-in route and an independent fallback. */
        public function __construct(
            private readonly PathMatcher $paths,
            private readonly RequestHandlerInterface $endpoint,
            private readonly RequestHandlerInterface $fallback,
        ) {
        }

        /** Select the handler before touching the session layer. */
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $handler = $this->paths->matches($request->getUri()->getPath()) ? $this->endpoint : $this->fallback;
            return $handler->handle($request);
        }
    };
};
