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

use Milpa\FormSessions\FormFlow;
use Milpa\FormSessions\FormSessionHandler;
use Milpa\FormSessions\InMemoryFormSessionStore;
use Milpa\FormSessions\SqliteFormSessionStore;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Create one lazy endpoint for routes.php. Explicit null selects process-local storage.
 * The definition, business callback and owner resolver must be safe to reuse across requests.
 *
 * @param Closure(): FormFlow                                                      $define
 * @param callable(array<string, array<string, mixed>>, string): ResponseInterface $onCommit
 * @param null|callable(ServerRequestInterface): mixed                             $ownerScope
 *
 * @return Closure(): RequestHandlerInterface
 */
return static function (
    Closure $define,
    ClockInterface $clock,
    ResponseFactoryInterface $responses,
    callable $onCommit,
    ?string $sqlitePath,
    ?callable $ownerScope = null,
): Closure {
    return static function () use ($define, $clock, $responses, $onCommit, $sqlitePath, $ownerScope): RequestHandlerInterface {
        static $handler;
        return $handler ??= new FormSessionHandler(
            $define(),
            $sqlitePath === null
                ? new InMemoryFormSessionStore($clock)
                : new SqliteFormSessionStore($sqlitePath, $clock),
            $responses,
            $onCommit,
            $ownerScope,
        );
    };
};
