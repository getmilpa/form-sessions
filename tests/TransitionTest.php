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

use Milpa\FormSessions\FormSessionConflict;
use Milpa\FormSessions\FormSessionHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/** Observable ordering, owner isolation, localized validation and final effects. */
final class TransitionTest extends WebCase
{
    /** The explicit confirmation delivers typed values and consumes the draft once. */
    public function testFinalPostCallsBusinessOnceWithTypedAnswers(): void
    {
        $review = $this->ready();
        self::assertSame([], $this->records);
        $this->send('POST', $review, status: 201);
        self::assertSame([$review['_draft']], $this->ids);
        self::assertSame([['who' => ['name' => 'Ada'], 'plan' => ['count' => 3], 'when' => ['days' => 4]]], $this->records);
        $this->send('POST', $review, status: 409);
        $this->send('GET', ['_draft' => $review['_draft']], status: 409);
        self::assertCount(1, $this->records);
    }

    /** An invalid field may change the HTML for this response only. */
    public function testInvalidInputPreservesRevisionAndEscapesLocalizedAlert(): void
    {
        $first = $this->first();
        $response = $this->send('POST', $first + ['name' => '<'], status: 422, locale: 'es-MX;q=1,en');
        $html = (string) $response->getBody();
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Name &lt;test&gt;', $html);
        self::assertStringContainsString('demasiado corto', $html);
        self::assertStringContainsString('value="&lt;"', $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('Continuar', $html);
        self::assertStringNotContainsString('<test>', $html);
        self::assertSame($first, self::controls($response, 'who'));
        $next = $this->send('POST', $first + ['name' => 'Ada <script>']);
        self::assertStringNotContainsString('Ada', (string) $next->getBody());
        self::assertNotSame($first['_token'], self::controls($next, 'plan')['_token']);
        $edit = $this->send('GET', ['_draft' => $first['_draft'], '_step' => 'who']);
        self::assertStringContainsString('Ada &lt;script&gt;', (string) $edit->getBody());
    }

    /** Only completed names and the next step can be addressed. */
    public function testCannotSkipOrConfirmAnIncompletePrefix(): void
    {
        $first = $this->first();
        foreach (['plan', 'when', 'missing', '@commit'] as $name) {
            $this->send('GET', ['_draft' => $first['_draft'], '_step' => $name], status: 409);
            $this->send('POST', ['_step' => $name] + $first, status: 409);
        }
        self::assertSame([], $this->records);
        self::assertSame($first, self::controls($this->send('GET', ['_draft' => $first['_draft']]), 'who'));
    }

    /** Refuse answers from other pages even if the current answer is valid. */
    public function testRejectsClientHistoryAndControlOverrides(): void
    {
        $first = $this->first();
        $second = self::controls($this->send('POST', $first + ['name' => 'Ada']), 'plan');
        foreach (['name', 'ownerScope', 'milpa.session_id', 'steps', '_other', 'days', 22] as $key) {
            $this->send('POST', $second + ['count' => 2, $key => 'New'], status: 409);
        }
        $third = self::controls($this->send('POST', $second + ['count' => 2]), 'when');
        $review = self::controls($this->send('POST', $third + ['days' => 3]), '@commit');
        $this->send('POST', $review + ['count' => '6'], status: 409);
        $this->send('POST', $review, status: 201);
        self::assertSame('Ada', $this->records[0]['who']['name']);
        self::assertSame(2, $this->records[0]['plan']['count']);
    }

    /** A rejected replacement leaves the original confirmation usable. */
    public function testRejectedEditPreservesEveryCompletedStep(): void
    {
        $review = $this->ready();
        $edit = self::controls($this->send('GET', ['_draft' => $review['_draft'], '_step' => 'plan']), 'plan');
        $error = $this->send('POST', $edit + ['count' => '12'], status: 422);
        self::assertSame($edit, self::controls($error, 'plan'));
        self::assertSame($review, self::controls($this->send('GET', ['_draft' => $review['_draft']]), '@commit'));
        $this->send('POST', $review, status: 201);
        self::assertSame(3, $this->records[0]['plan']['count']);
    }

    /** A valid edit invalidates every dependent answer and old confirmation. */
    public function testEditTruncatesSuffixAndRequiresNewConfirmation(): void
    {
        $review = $this->ready();
        $edit = self::controls($this->send('GET', ['_draft' => $review['_draft'], '_step' => 'who']), 'who');
        $second = self::controls($this->send('POST', $edit + ['name' => 'Grace']), 'plan');
        $this->send('POST', $review, status: 409);
        $this->send('POST', ['_step' => '@commit'] + $second, status: 409);
        $this->send('POST', ['_step' => 'when', 'days' => 2] + $second, status: 409);
        self::assertSame([], $this->records);
        $third = self::controls($this->send('POST', $second + ['count' => 5]), 'when');
        $again = self::controls($this->send('POST', $third + ['days' => 1]), '@commit');
        $this->send('POST', $again, status: 201);
        self::assertSame([['who' => ['name' => 'Grace'], 'plan' => ['count' => 5], 'when' => ['days' => 1]]], $this->records);
    }

    /** The last successful write invalidates every older tab. */
    public function testStaleTabCannotReplaceFirstAnswer(): void
    {
        $first = $this->first();
        $second = self::controls($this->send('POST', $first + ['name' => 'Ada']), 'plan');
        $this->send('POST', $first + ['name' => 'Old'], status: 409);
        $this->send('POST', ['_token' => 'wrong'] + $second + ['count' => 3], status: 409);
        self::assertSame($second, self::controls($this->send('GET', ['_draft' => $first['_draft']]), 'plan'));
    }

    /** A draft ID and token alone never grant access across scopes. */
    public function testFlowAndOwnerBindAllOperations(): void
    {
        $first = $this->first();
        $other = $this->endpoint(self::flow(id: 'grant'));
        $this->send('GET', ['_draft' => $first['_draft']], 'owner-b', status: 409);
        $this->send('POST', $first + ['name' => 'Eve'], 'owner-b', status: 409);
        $this->send('POST', $first + ['name' => 'Eve'], handler: $other, status: 409);
        $review = $this->ready();
        $this->send('GET', ['_draft' => $review['_draft'], '_step' => 'who'], 'owner-b', status: 409);
        $this->send('POST', $review, 'owner-b', status: 409);
        $this->send('POST', $review, handler: $other, status: 409);
        self::assertSame([], $this->records);
        $this->send('POST', $review, status: 201);
    }

    /** An earlier field can become invalid before the next screen is submitted. */
    public function testRevalidatesRetainedPrefixOnEachPost(): void
    {
        $second = self::controls($this->send('POST', $this->first() + ['name' => 'Ada']), 'plan');
        $changed = $this->endpoint(self::flow(min: 4));
        $error = $this->send('POST', $second + ['count' => 2], handler: $changed, status: 422);
        self::assertSame($second['_token'], self::controls($error, 'who')['_token']);
        self::assertSame($second, self::controls($this->send('GET', ['_draft' => $second['_draft']]), 'plan'));
    }

    /**
     * Tighten exactly one declared constraint at a time.
     *
     * @return iterable<string, array{int, int, int, string}>
     */
    public static function revisions(): iterable
    {
        yield 'first' => [4, 8, 1, 'who'];
        yield 'second' => [2, 2, 1, 'plan'];
        yield 'last' => [2, 8, 5, 'when'];
    }

    /** Every stored answer must satisfy the current schema at confirmation. */
    #[DataProvider('revisions')]
    public function testFinalRevalidatesEveryStep(int $min, int $limit, int $last, string $which): void
    {
        $review = $this->ready();
        $current = $this->endpoint(self::flow($min, $limit, $last));
        $error = $this->send('POST', $review, handler: $current, status: 422);
        self::assertSame($review['_token'], self::controls($error, $which)['_token']);
        self::assertSame([], $this->records);
        $this->send('POST', $review, status: 201);
    }

    /** Reading or editing near expiry cannot extend the original deadline. */
    public function testDeadlineIsAbsoluteAndInclusive(): void
    {
        $first = $this->first();
        $review = $this->ready();
        $this->time->second += 1799;
        $update = self::controls($this->send('POST', $first + ['name' => 'Ada']), 'plan');
        $this->time->second++;
        $this->send('GET', ['_draft' => $review['_draft']], status: 409);
        $this->send('POST', $update + ['count' => 2], status: 409);
        $this->send('POST', $review, status: 409);
        self::assertSame([], $this->records);
    }

    /** A business exception propagates even when its type matches a navigation refusal. */
    public function testCallbackExceptionIsPropagatedAndNeverRetried(): void
    {
        $calls = 0;
        $failure = new FormSessionConflict();
        $callback = static function () use (&$calls, $failure): ResponseInterface {
            $calls++;
            throw $failure;
        };
        $handler = new FormSessionHandler(self::flow(), $this->store, $this->factory, $callback);
        $review = $this->ready();
        try {
            $this->send('POST', $review, handler: $handler);
            self::fail('The business exception was swallowed.');
        } catch (FormSessionConflict $actual) {
            self::assertSame($failure, $actual);
        }
        $this->send('POST', $review, handler: $handler, status: 409);
        self::assertSame(1, $calls);
    }
}
