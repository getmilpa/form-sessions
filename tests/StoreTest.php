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

use Milpa\FormSessions\FormDraft;
use Milpa\FormSessions\FormSessionConflict;
use Milpa\FormSessions\InMemoryFormSessionStore;
use PHPUnit\Framework\Attributes\DataProvider;

/** Common invariants for the process-local and cross-process stores. */
final class StoreTest extends StorageCase
{
    /** Require both flow and exact owner in addition to the ID. */
    #[DataProvider('adapters')]
    public function testStrictScopeAndFlow(bool $sqlite): void
    {
        $store = $this->adapter($sqlite);
        $draft = $store->start(self::flow(), 'Alice');
        self::assertEquals($draft, $store->read('join', 'Alice', $draft->id));
        self::assertNotSame('Alice', $draft->ownerHash);
        self::refused(fn () => $store->read('grant', 'Alice', $draft->id));
        self::refused(fn () => $store->read('join', 'alice', $draft->id));
        self::refused(fn () => $store->read('join', 'Alice', ''));
        self::refused(fn () => $store->read('join', 'Alice', str_repeat('z', 32)));
    }

    /** Move the clock back after expiry to distinguish deletion from a hidden row. */
    #[DataProvider('adapters')]
    public function testHardDeadlinePurgesAndFreesCapacity(bool $sqlite): void
    {
        $store = $this->adapter($sqlite, 1);
        $draft = $store->start(self::flow(), 'Alice');
        self::assertSame($this->time->second + 1800, $draft->expiresAt);
        $this->time->second += 1799;
        $new = $store->save($draft, ['who' => ['name' => 'Ada']]);
        self::assertSame($draft->expiresAt, $new->expiresAt);
        self::refused(fn () => $store->start(self::flow(), 'Bob'));
        $this->time->second++;
        self::refused(fn () => $store->read('join', 'Alice', $draft->id));
        $this->time->second--;
        self::refused(fn () => $store->read('join', 'Alice', $draft->id));
        self::assertNotSame($draft->id, $store->start(self::flow(), 'Bob')->id);
    }

    /** Recheck expiry on write even if the preceding read was valid. */
    #[DataProvider('adapters')]
    public function testExpiryBetweenValidationAndReservation(bool $sqlite): void
    {
        $store = $this->adapter($sqlite);
        $a = $store->start(self::flow(), 'owner');
        $b = $store->start(self::flow(), 'owner');
        $this->time->second = $a->expiresAt;
        self::refused(fn () => $store->claim($a));
        self::refused(fn () => $store->save($b, ['who' => ['name' => 'Ada']]));
    }

    /** Reject stale transitions and retain no answers in the claim. */
    #[DataProvider('adapters')]
    public function testOnlyLatestSnapshotCanWriteOrClaim(bool $sqlite): void
    {
        $store = $this->adapter($sqlite);
        $first = $store->start(self::flow(), 'owner');
        $next = $store->save($first, ['data' => ['a' => true, 'b' => 3.0, 'c' => 'á', 'd' => 1]]);
        self::assertNotSame($first->token, $next->token);
        self::assertSame($next->steps, $store->read('join', 'owner', $first->id)->steps);
        self::refused(fn () => $store->save($first, []));
        self::refused(fn () => $store->claim($first));
        $changed = new FormDraft($next->id, $next->flowId, $next->ownerHash, $next->expiresAt, $next->token);
        self::refused(fn () => $store->claim($changed));
        $claim = $store->claim($next);
        self::assertSame([], $claim->steps);
        self::assertSame('committing', $claim->state);
        self::assertNotSame($next->token, $claim->token);
        self::refused(fn () => $store->claim($next));
        self::refused(fn () => $store->save($next, []));
        self::refused(fn () => $store->claim($claim));
        self::refused(fn () => $store->save($claim, []));
        self::refused(fn () => $store->read('join', 'owner', $first->id));
        $store->finish($claim, true);
        self::refused(fn () => $store->read('join', 'owner', $first->id));
    }

    /** Outcomes occupy a slot until expiry and cannot replace newer drafts. */
    #[DataProvider('adapters')]
    public function testTerminalMarkersCountUntilDeadline(bool $sqlite): void
    {
        $store = $this->adapter($sqlite, 1);
        $first = $store->start(self::flow(), 'a');
        $store->finish($first, true);
        $claim = $store->claim($first);
        $store->finish($claim, false);
        self::refused(fn () => $store->start(self::flow(), 'b'));
        $this->time->second = $first->expiresAt;
        $other = $store->start(self::flow(), 'b');
        $store->finish($claim, true);
        self::assertEquals($other, $store->read('join', 'b', $other->id));
        self::refused(fn () => $store->claim($first));
    }

    /**
     * Include identity strings that would otherwise normalize or truncate.
     *
     * @return iterable<array{string}>
     */
    public static function badScopes(): iterable
    {
        foreach (['', ' ', ' a', "b\n", "a\0b", str_repeat('a', 257)] as $input) {
            yield [$input];
        }
    }

    /** A missing or ambiguous identity cannot create a draft. */
    #[DataProvider('badScopes')]
    public function testRejectsUnusableIdentity(string $bad): void
    {
        $this->expectException(FormSessionConflict::class);
        $this->store->start(self::flow(), $bad);
    }

    /** A capacity outside the documented bounds is a programming error. */
    public function testRefusesInvalidCapacity(): void
    {
        foreach ([0, -1, 100001] as $n) {
            try {
                new InMemoryFormSessionStore($this->time, $n);
                self::fail('Accepted invalid capacity');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('Capacity', $error->getMessage());
            }
        }
    }

    /** Exercise the collision branch without weakening random ID generation. */
    public function testInsertDoesNotOverwriteAnId(): void
    {
        $store = new InMemoryFormSessionStore($this->time);
        $draft = $store->start(self::flow(), 'a');
        $insert = new \ReflectionMethod($store, 'insert');
        self::refused(fn () => $insert->invoke($store, $draft->revision('failed')));
        self::assertSame($draft, $store->read('join', 'a', $draft->id));
    }
}
