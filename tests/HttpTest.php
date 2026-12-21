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

use Milpa\Command\Operation;
use Milpa\FormSessions\FormFlow;
use Milpa\FormSessions\FormSessionHandler;
use Milpa\FormSessions\FormStep;
use Milpa\WebSecurity\CsrfMiddleware;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

/** Structural and application boundaries of the endpoint. */
final class HttpTest extends WebCase
{
    /** Check both the HTTP status and the allow-list returned to the client. */
    public function testMethodPolicy(): void
    {
        foreach (['DELETE', 'HEAD', 'PUT', 'OPTIONS', 'PATCH'] as $method) {
            $response = $this->send($method, status: 405);
            self::assertSame('GET, POST', $response->getHeaderLine('Allow'));
        }
    }

    /** Session and CSRF attributes must originate upstream. */
    public function testRequiresTrustedAttributesAndLocalAction(): void
    {
        $raw = new ServerRequest('GET', '/join');
        $csrf = $raw->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'token');
        $owner = $raw->withAttribute('milpa.session_id', 'a');
        $unsafe = $owner->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, '  ');
        $empty = new ServerRequest('GET', '');
        $empty = $empty->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 't')->withAttribute('milpa.session_id', 'a');
        foreach ([$raw, $csrf, $owner, $unsafe, $empty] as $request) {
            self::assertSame(403, $this->handler->handle($request)->getStatusCode());
        }
    }

    /** A trusted owner resolver can deny an existing session or select a stable identity. */
    public function testExplicitOwnerResolver(): void
    {
        $custom = new FormSessionHandler(
            self::flow(),
            $this->store,
            $this->factory,
            $this->record(...),
            static fn (ServerRequestInterface $r): mixed => $r->getAttribute('account'),
        );
        $this->send('GET', handler: $custom, status: 403);
        $request = (new ServerRequest('GET', '/join'))->withAttribute('account', 'a')
            ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'csrf');
        $first = self::controls($custom->handle($request), 'who');
        $post = $request->withMethod('POST')->withParsedBody($first + ['name' => 'Ada']);
        self::assertSame(409, $custom->handle($post->withAttribute('account', 'b'))->getStatusCode());
        self::assertSame(200, $custom->handle($post)->getStatusCode());
    }

    /** Explicit navigation controls cannot start a new draft. */
    public function testMalformedQueries(): void
    {
        $first = $this->first();
        foreach ([['_token' => 'stale'], ['_step' => 'who'], ['_draft' => []], ['_draft' => ''], ['_draft' => $first['_draft'], '_step' => []]] as $bad) {
            $this->send('GET', $bad, status: 409);
        }
    }

    /** A query string or an unread body cannot supply step credentials. */
    public function testOnlyParsedBodies(): void
    {
        $post = (new ServerRequest('POST', '/join'))->withAttribute('milpa.session_id', 'owner-a')
            ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'valid')->withQueryParams($this->first());
        foreach ([null, new \stdClass(), []] as $body) {
            self::assertSame(409, $this->handler->handle($post->withParsedBody($body))->getStatusCode());
        }
    }

    /** Empty, missing and shaped controls must all leave the draft unmodified. */
    public function testInvalidControls(): void
    {
        $first = $this->first();
        foreach (['_draft', '_token', '_step'] as $key) {
            foreach (['', [], 123, null] as $bad) {
                $this->send('POST', [$key => $bad] + $first, status: 409);
            }
            $this->send('POST', array_diff_key($first, [$key => true]), status: 409);
        }
        self::assertSame($first, self::controls($this->send('GET', ['_draft' => $first['_draft']]), 'who'));
    }

    /** Reject shaped or non-representable field values without disclosing them. */
    public function testMalformedKnownFieldsReturnLocalizedErrors(): void
    {
        $one = $this->first();
        $reply = $this->send('POST', $one + ['name' => ['marker']], status: 422, locale: 'es');
        self::assertSame($one, self::controls($reply, 'who'));
        self::assertStringContainsString('Valor no válido.', (string) $reply->getBody());
        self::assertStringNotContainsString('marker', (string) $reply->getBody());
        $next = $this->send('POST', $one + ['name' => '9223372036854775808']);
        $other = new FormFlow('join', [self::step('who', 'name', ['type' => 'integer']), self::flow()->step('plan')]);
        $field = $this->send('GET', ['_draft' => $one['_draft'], '_step' => 'who'], handler: $this->endpoint($other), status: 422);
        self::assertStringContainsString('Invalid value.', (string) $field->getBody());
        $this->send('POST', self::controls($next, 'plan') + ['count' => 2], handler: $this->endpoint($other), status: 422);
    }

    /** Bound the encoded size of the whole prefix, including container names. */
    public function testCumulativeLimitAndRetry(): void
    {
        $this->handler = $this->endpoint(new FormFlow('join', [
            self::flow()->step('who'),
            self::step('job', 'role', ['type' => 'string']),
        ], maxBytes: 256));
        $one = $this->first();
        $this->send('POST', $one + ['name' => str_repeat('ñ', 128)], status: 413);
        $two = self::controls($this->send('POST', $one + ['name' => str_repeat('a', 140)]), 'job');
        $this->send('POST', $two + ['role' => str_repeat('b', 140)], status: 413);
        $review = $this->send('POST', $two + ['role' => 'Tutor'], locale: 'es');
        self::assertStringContainsString('Confirmar', (string) $review->getBody());
        self::assertStringNotContainsString('Tutor', (string) $review->getBody());
        $this->send('POST', self::controls($review, '@commit'), status: 201);
    }

    /** Defaults, omissions and scalar conversions must agree at submission and confirmation. */
    public function testSingleStepUsesOriginalFieldInputs(): void
    {
        $operation = new Operation('quote', 'Quote', self::unused(...), [
            'type' => 'object',
            'properties' => [
                'option' => ['type' => 'boolean'],
                'rate' => ['type' => 'number'],
                'amount' => ['type' => 'integer', 'default' => 4],
                'note' => ['type' => 'string'],
            ],
        ]);
        $this->handler = $this->endpoint(new FormFlow('join', [new FormStep('who', $operation)]));
        $first = $this->first();
        $this->send('POST', $first + ['rate' => '1e999'], status: 422);
        $this->send('POST', $first + ['rate' => 'invalid'], status: 422);
        $review = self::controls($this->send('POST', $first + ['option' => 'on', 'rate' => '2.5']), '@commit');
        $this->send('POST', $review, status: 201);
        self::assertSame(['option' => true, 'rate' => 2.5, 'amount' => 4, 'note' => null], $this->records[0]['who']);
    }
}
