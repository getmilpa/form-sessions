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
use Milpa\FormSessions\FormSessionStoreInterface;
use Milpa\FormSessions\FormStep;
use Milpa\FormSessions\InMemoryFormSessionStore;
use Milpa\WebSecurity\CsrfMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Exercise the public handler using only HTML controls and PSR-7 requests. */
abstract class WebCase extends TestCase
{
    protected ManualClock $time;
    protected Psr17Factory $factory;
    protected FormSessionStoreInterface $store;
    protected FormSessionHandler $handler;
    /** @var list<array<string, array<string, mixed>>> */
    protected array $records = [];
    /** @var list<string> */
    protected array $ids = [];

    /** Each test starts without any stored answer. */
    protected function setUp(): void
    {
        $this->time = new ManualClock();
        $this->factory = new Psr17Factory();
        $this->store = new InMemoryFormSessionStore($this->time);
        $this->handler = $this->endpoint();
    }

    /** An Operation describes fields. Its own effect must never run here. */
    public static function unused(): never
    {
        throw new \LogicException('Unexpected Operation dispatch.');
    }

    /** Return a three-step flow with independently adjustable constraints. */
    protected static function flow(int $min = 2, int $limit = 8, int $last = 1, string $id = 'join'): FormFlow
    {
        return new FormFlow($id, [
            self::step('who', 'name', ['type' => 'string', 'minLength' => $min, 'description' => 'Name <test>']),
            self::step('plan', 'count', ['type' => 'integer', 'maximum' => $limit]),
            self::step('when', 'days', ['type' => 'integer', 'minimum' => $last]),
        ]);
    }

    /**
     * Define one required scalar field on a public Operation.
     *
     * @param array<string, mixed> $rules
     */
    protected static function step(string $name, string $field, array $rules): FormStep
    {
        return new FormStep($name, new Operation($name, 'Test registration', self::unused(...), [
            'type' => 'object',
            'properties' => [$field => $rules],
            'required' => [$field],
        ]));
    }

    /** Build the endpoint against the current store, recording only actual business effects. */
    protected function endpoint(?FormFlow $flow = null): FormSessionHandler
    {
        return new FormSessionHandler($flow ?? self::flow(), $this->store, $this->factory, $this->record(...));
    }

    /**
     * Record the actual typed values and ID, independently of the HTTP status.
     *
     * @param array<string, array<string, mixed>> $values
     */
    public function record(array $values, string $id): ResponseInterface
    {
        $this->records[] = $values;
        $this->ids[] = $id;
        return $this->factory->createResponse(201);
    }

    /**
     * Simulate upstream session and CSRF attributes for handler-only tests.
     *
     * @param array<mixed> $input
     */
    protected function send(
        string $method,
        array $input = [],
        string $owner = 'owner-a',
        ?RequestHandlerInterface $handler = null,
        int $status = 200,
        string $locale = 'en',
    ): ResponseInterface {
        $request = (new ServerRequest($method, '/join'))
            ->withAttribute('milpa.session_id', $owner)
            ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'token<&>')
            ->withHeader('Accept-Language', $locale);
        $req = $method === 'GET' ? $request->withQueryParams($input) : $request->withParsedBody($input);
        $response = ($handler ?? $this->handler)->handle($req);
        self::assertSame($status, $response->getStatusCode(), $method . ' ' . (string) $response->getBody());
        return $response;
    }

    /**
     * Extract values a browser would submit from the rendered form.
     *
     * @return array<string, string>
     */
    protected static function controls(ResponseInterface $response, string $step): array
    {
        $html = (string) $response->getBody();
        self::assertSame(1, substr_count($html, '<form '));
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $html, $matches, PREG_SET_ORDER);
        self::assertCount(4, $matches);
        $result = [];
        foreach ($matches as $match) {
            $result[$match[1]] = html_entity_decode($match[2], ENT_QUOTES);
        }
        self::assertSame($step, $result['_step']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $result['_draft']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $result['_token']);
        self::assertNotSame($result['_draft'], $result['_token']);
        self::assertNotEmpty($result['_csrf']);
        return $result;
    }

    /**
     * Begin a registration.
     *
     * @return array<string, string>
     */
    protected function first(): array
    {
        return self::controls($this->send('GET'), 'who');
    }

    /**
     * Complete every step, leaving the business effect pending.
     *
     * @return array<string, string>
     */
    protected function ready(): array
    {
        $second = self::controls($this->send('POST', $this->first() + ['name' => 'Ada']), 'plan');
        $third = self::controls($this->send('POST', $second + ['count' => '3']), 'when');
        return self::controls($this->send('POST', $third + ['days' => '4']), '@commit');
    }
}
