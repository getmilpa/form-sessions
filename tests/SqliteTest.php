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

use Milpa\FormSessions\FormSessionHandler;
use Milpa\FormSessions\SqliteFormSessionStore;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/** Verify SQLite state independently using a second connection. */
final class SqliteTest extends StorageCase
{
    private function database(): PDO
    {
        return new PDO('sqlite:' . $this->path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function scalar(string $expression): mixed
    {
        $statement = $this->database()->prepare($expression);
        $statement->execute();
        return $statement->fetchColumn();
    }

    /** Observe the reservation from a separate connection before recording success. */
    public function testLazyWalAndDurableReservation(): void
    {
        $a = $this->adapter(true);
        $b = $this->adapter(true);
        self::assertSame([], glob($this->dir . '/*'));
        $draft = $a->start(self::flow(), 'owner');
        self::assertFileExists($this->path . '-wal');
        self::assertSame('wal', $this->scalar('PRAGMA journal_mode'));
        $saved = $b->save($draft, ['who' => ['name' => 'Ada']]);
        $visible = $a->read('join', 'owner', $draft->id);
        self::assertEquals($saved, $visible);
        $claim = $a->claim($visible);
        self::assertSame('committing', $this->scalar('SELECT state FROM milpa_form_sessions'));
        self::assertSame('[]', $this->scalar('SELECT payload FROM milpa_form_sessions'));
        self::refused(fn () => $b->claim($saved));
        self::refused(fn () => $b->save($saved, []));
        $a->finish($claim, true);
        $b->finish($claim, false);
        self::assertSame('committed', $this->scalar('SELECT state FROM milpa_form_sessions'));
    }

    /** A second writer must already be excluded when the clock is read. */
    public function testClockRunsInsideImmediateTransaction(): void
    {
        $this->adapter(true)->start(self::flow(), 'a');
        $db = $this->database();
        $db->exec('PRAGMA busy_timeout = 1');
        $clock = new class ($db) implements ClockInterface {
            public int $blocked = 0;

            public function __construct(private PDO $db)
            {
            }

            public function now(): \DateTimeImmutable
            {
                try {
                    $this->db->exec('BEGIN IMMEDIATE');
                    $this->db->exec('ROLLBACK');
                } catch (\PDOException $failure) {
                    if (($failure->errorInfo[1] ?? null) === 5) {
                        $this->blocked++;
                    }
                }
                return new \DateTimeImmutable('@1700000000');
            }
        };
        $store = new SqliteFormSessionStore($this->path, $clock, busyTimeoutMs: 10);
        $draft = $store->start(self::flow(), 'b');
        $store->read('join', 'b', $draft->id);
        $store->claim($draft);
        self::assertSame(3, $clock->blocked);
    }

    /** Database contention before reservation must leave the callback untouched. */
    public function testBusyWriterCannotInvokeBusiness(): void
    {
        $this->store = new SqliteFormSessionStore($this->path, $this->time, busyTimeoutMs: 5);
        $this->handler = $this->endpoint();
        $review = $this->ready();
        $db = $this->database();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $this->send('POST', $review);
            self::fail('Expected a busy write lock');
        } catch (\PDOException $error) {
            self::assertSame(5, $error->errorInfo[1] ?? null);
        } finally {
            $db->exec('ROLLBACK');
        }
        self::assertSame([], $this->records);
        $this->send('POST', $review, status: 201);
    }

    /** A throwing callback leaves a persistent failure marker across store instances. */
    public function testFailureLeavesTerminalRecordAndNoAutomaticRetry(): void
    {
        $this->store = $this->adapter(true);
        $this->handler = $this->endpoint();
        $review = $this->ready();
        $calls = 0;
        $callback = function () use (&$calls): ResponseInterface {
            $calls++;
            self::assertSame('committing', $this->scalar('SELECT state FROM milpa_form_sessions'));
            throw new \DomainException('Business failure');
        };
        $handler = new FormSessionHandler(self::flow(), $this->store, $this->factory, $callback);
        try {
            $this->send('POST', $review, handler: $handler);
            self::fail('Expected a business failure');
        } catch (\DomainException $error) {
            self::assertSame('Business failure', $error->getMessage());
        }
        self::assertSame('failed', $this->scalar('SELECT state FROM milpa_form_sessions'));
        $this->store = $this->adapter(true);
        $this->send('POST', $review, handler: $this->endpoint(), status: 409);
        self::assertSame(1, $calls);
    }

    /** If settlement fails, the committed reservation still excludes a second effect. */
    public function testFailureToPersistSuccessCannotReopenAClaim(): void
    {
        $this->store = $this->adapter(true);
        $this->handler = $this->endpoint();
        $review = $this->ready();
        $this->database()->exec(<<<'SQL'
            CREATE TRIGGER no_finish BEFORE UPDATE ON milpa_form_sessions
            WHEN NEW.state = 'committed' BEGIN SELECT RAISE(ABORT, 'storage failure'); END
            SQL);
        try {
            $this->send('POST', $review);
            self::fail('Expected a settlement failure');
        } catch (\PDOException $error) {
            self::assertStringContainsString('storage failure', $error->getMessage());
        }
        self::assertSame('committing', $this->scalar('SELECT state FROM milpa_form_sessions'));
        $this->send('POST', $review, status: 409);
        self::assertCount(1, $this->records);
    }

    /**
     * Use actual SQLite triggers to interrupt or ignore a write.
     *
     * @return iterable<string, array{string}>
     */
    public static function failures(): iterable
    {
        yield 'ignored write' => ['IGNORE'];
        yield 'automatic rollback' => ["ROLLBACK, 'rejected'"];
        yield 'failed write' => ["ABORT, 'aborted'"];
    }

    /** The effect cannot start before a verified, durable reservation. */
    #[DataProvider('failures')]
    public function testUnwrittenReservationNeverDispatches(string $fault): void
    {
        $this->store = $this->adapter(true);
        $this->handler = $this->endpoint();
        $review = $this->ready();
        $db = $this->database();
        $db->exec("CREATE TRIGGER fault BEFORE UPDATE ON milpa_form_sessions BEGIN SELECT RAISE({$fault}); END");
        try {
            $this->send('POST', $review);
            self::fail('Expected reservation failure');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($fault === 'IGNORE' ? 'persist' : 'SQLSTATE', $error->getMessage());
        }
        self::assertSame('open', $this->scalar('SELECT state FROM milpa_form_sessions'));
        self::assertSame([], $this->records);
        $db->exec('DROP TRIGGER fault');
        $this->send('POST', $review, status: 201);
    }

    /** An expired claim remains consumed even after a long callback finishes. */
    public function testLateSettlementCannotResurrectAnExpiredDraft(): void
    {
        $this->store = $this->adapter(true);
        $this->handler = $this->endpoint();
        $review = $this->ready();
        $handler = new FormSessionHandler(self::flow(), $this->store, $this->factory, function (): ResponseInterface {
            $this->time->second += 1800;
            return $this->factory->createResponse(201);
        });
        $this->send('POST', $review, handler: $handler, status: 201);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM milpa_form_sessions'));
        $this->send('POST', $review, status: 409);
    }

    /** Invalid stored JSON cannot be treated as an empty form. */
    public function testCorruptPayloadFailsClosed(): void
    {
        $store = $this->adapter(true);
        $draft = $store->start(self::flow(), 'a');
        $this->database()->exec("UPDATE milpa_form_sessions SET payload = 'invalid'");
        $this->expectException(\JsonException::class);
        $store->read('join', 'a', $draft->id);
    }

    /**
     * Cover non-file destinations and timeout bounds.
     *
     * @return iterable<array{string,int}>
     */
    public static function invalid(): iterable
    {
        foreach (['', 'relative', ':memory:', '/a/', '/a/../b', '/./a', "/a\0", ' /a', '/a ', '//x'] as $bad) {
            yield [$bad, 10];
        }
        yield ['/x', 0];
        yield ['/x', 60001];
    }

    /** Configuration failures precede all filesystem access. */
    #[DataProvider('invalid')]
    public function testInvalidOptions(string $path, int $timeout): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqliteFormSessionStore($path, $this->time, busyTimeoutMs: $timeout);
    }
}
